<?php

declare(strict_types=1);

namespace App\Services\Procurement\Prepare;

use App\Dto\Procurement\Prepare\Archive\ArchiveBudget;
use App\Dto\Procurement\Prepare\Archive\ArchiveEntry;
use App\Dto\Procurement\Prepare\Gsfx\GsfxChapter;
use App\Dto\Procurement\Prepare\Gsfx\GsfxDocument;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Enums\Procurement\Document\ArchiveViolation;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Exceptions\Procurement\Prepare\ToolCleanupUnconfirmed;
use App\Exceptions\Procurement\Prepare\ToolFailed;
use App\Exceptions\Procurement\Prepare\ToolUnavailable;
use App\Services\Procurement\Prepare\Archive\ArchiveEntryValidator;
use App\Services\Procurement\Prepare\Archive\ArchiveExtractor;
use App\Services\Procurement\Prepare\Archive\ArchiveValidationException;
use App\Services\Procurement\Prepare\Archive\ArchiveWorkspaceHelper;
use App\Services\Procurement\Prepare\Arps\Arps110Parser;
use App\Services\Procurement\Prepare\Gge\GgeXmlParser;
use App\Services\Procurement\Prepare\Gsfx\GsfxCoreReader;
use App\Services\Procurement\Prepare\Gsfx\GsfxReader;
use App\Services\Procurement\Prepare\Gsfx\GsfxUnreadableException;
use App\Services\Procurement\Prepare\Tools\BoundedToolProcess;
use App\Services\Procurement\Prepare\Tools\GenericXmlTextExtractor;
use App\Services\Procurement\Prepare\Tools\IsolatedPhpRunner;
use App\Services\Procurement\Prepare\Tools\OfficeObjects;
use App\Support\Config\TypedConfig;
use App\Support\Files\PipelineTemporaryFile;
use App\Support\Numbers\DecimalNormalizer;
use App\Support\Time\Monotonic;
use RuntimeException;

/**
 * Shared deterministic native estimate parser for `.gsfx`, `.gge`, `.xml` (ГГЭ/ГрандСмета), and `.arps`.
 */
final readonly class NativeEstimateParser
{
    public function __construct(
        private ArchiveExtractor $extractor,
        private ArchiveEntryValidator $entryValidator,
        private NativeEstimateFormatDetector $detector = new NativeEstimateFormatDetector,
        private GgeXmlParser $ggeParser = new GgeXmlParser,
        private Arps110Parser $arpsParser = new Arps110Parser,
        private GsfxReader $gsfxReader = new GsfxReader,
        private ?BoundedToolProcess $tools = null,
        private GenericXmlTextExtractor $genericXmlExtractor = new GenericXmlTextExtractor,
    ) {}

    /**
     * @return array{
     *     tool: string,
     *     kind: RepresentationKind,
     *     json: string,
     *     text: string,
     *     sections: int,
     *     positions: int,
     *     meta: array<string, mixed>,
     *     entries: list<ArchiveEntry>,
     *     budget: ?ArchiveBudget
     * }
     */
    public function parseLocal(string $localPath, string $extension, ?ArchiveBudget $budget = null, ?float $deadlineAt = null, ?ExecutionContext $execution = null): array
    {
        if ($extension === 'gsfx') {
            return $this->parseGsfx($localPath, $budget, $deadlineAt, $execution);
        }

        $detected = $this->detector->detect($localPath);
        if ($detected === null) {
            if (strtolower($extension) === 'xml') {
                return $this->parseGenericXml($localPath);
            }

            throw new RuntimeException('Неизвестный или неподдерживаемый нативный формат сметы.');
        }

        if ($detected === 'arps_1_10') {
            $parsed = $this->arpsParser->parse($localPath);
            $json = json_encode($parsed, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);

            return [
                'tool' => 'arps-110-parser',
                'kind' => RepresentationKind::StructuredXml,
                'json' => $json,
                'text' => $this->renderArpsPreview($parsed),
                'sections' => count($parsed['sections']),
                'positions' => count($parsed['items']),
                'meta' => [
                    'tool' => 'arps-110-parser',
                    'sections' => count($parsed['sections']),
                    'positions' => count($parsed['items']),
                    'warnings' => $parsed['warnings'],
                ],
                'entries' => [],
                'budget' => null,
            ];
        }

        if ($detected === 'grand_smeta_xml') {
            $maxBytes = TypedConfig::positiveInt('ai.prepare.gsfx_max_core_xml_mb', 16) * 1024 * 1024;
            $size = @filesize($localPath);
            if (! is_int($size) || $size > $maxBytes) {
                throw new ArchiveValidationException('XML-смета превышает допустимый размер.', ArchiveViolation::ResourceLimit);
            }
            $xmlBytes = (string) file_get_contents($localPath);
            $dto = $this->gsfxReader->parse('', $xmlBytes);
            $json = json_encode(NativeDtoSerializer::encode($dto), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
            $positions = $this->countGsfxPositions($dto->chapters);

            $gsfxWarnings = $this->collectGsfxWarnings($dto->chapters);
            $meta = [
                'tool' => 'gsfx-reader',
                'xml_inventory' => XmlInventory::read($localPath),
                'program_version' => $dto->passport->program_version,
                'sections' => count($dto->chapters),
                'positions' => $positions,
                'unmapped' => $dto->unmapped,
            ];
            if ($gsfxWarnings !== []) {
                $meta['warnings'] = $gsfxWarnings;
            }

            return [
                'tool' => 'gsfx-reader',
                'kind' => RepresentationKind::StructuredXml,
                'json' => $json,
                'text' => $this->renderGsfxPreview($dto),
                'sections' => count($dto->chapters),
                'positions' => $positions,
                'meta' => $meta,
                'entries' => [],
                'budget' => null,
            ];
        }

        $parsed = $this->ggeParser->parse($localPath);
        $json = json_encode($parsed, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);

        return [
            'tool' => 'gge-xml-parser',
            'kind' => RepresentationKind::StructuredXml,
            'json' => $json,
            'text' => $this->renderGgePreview($parsed),
            'sections' => count($parsed['sections']),
            'positions' => count($parsed['items']),
            'meta' => [
                'tool' => 'gge-xml-parser',
                'xml_inventory' => XmlInventory::read($localPath),
                'schema_family' => $parsed['schema_family'],
                'schema_version' => $parsed['schema_version'],
                'guid' => $parsed['guid'],
                'sections' => count($parsed['sections']),
                'positions' => count($parsed['items']),
            ],
            'entries' => [],
            'budget' => null,
        ];
    }

    /**
     * @return array{
     *     tool: string,
     *     kind: RepresentationKind,
     *     json: string,
     *     text: string,
     *     sections: int,
     *     positions: int,
     *     meta: array<string, mixed>,
     *     entries: list<ArchiveEntry>,
     *     budget: ?ArchiveBudget
     * }
     */
    private function parseGenericXml(string $localPath): array
    {
        $maxBytes = TypedConfig::positiveInt('ai.prepare.gsfx_max_core_xml_mb', 16) * 1024 * 1024;
        $extracted = $this->genericXmlExtractor->extract($localPath, maxBytes: $maxBytes);

        if ($extracted['truncated'] || trim($extracted['text']) === '') {
            throw new RuntimeException('Общее XML-представление пусто или усечено.');
        }

        return [
            'tool' => 'generic-xml-text-extractor',
            'kind' => RepresentationKind::Text,
            'json' => '',
            'text' => $extracted['text'],
            'sections' => $extracted['sections'],
            'positions' => 0,
            'meta' => [
                'tool' => 'generic-xml-text-extractor',
                'xml_inventory' => XmlInventory::read($localPath),
                'xml_kind' => 'generic',
                'root_tag' => $extracted['root_tag'],
                'sections' => $extracted['sections'],
                'truncated' => $extracted['truncated'],
            ],
            'entries' => [],
            'budget' => null,
        ];
    }

    /**
     * @return array{
     *     tool: string,
     *     kind: RepresentationKind,
     *     json: string,
     *     text: string,
     *     sections: int,
     *     positions: int,
     *     meta: array<string, mixed>,
     *     entries: list<ArchiveEntry>,
     *     budget: ArchiveBudget
     * }
     */
    private function parseGsfx(string $localZip, ?ArchiveBudget $budget, ?float $deadlineAt, ?ExecutionContext $execution = null): array
    {
        $budget ??= ArchiveBudget::fromConfig();
        $archiveSize = @filesize($localZip);
        $entries = $this->entryValidator->validate(
            entries: $this->extractor->listEntries(
                archivePath: $localZip,
                format: 'zip',
                deadlineAt: $deadlineAt,
                maxEntries: $budget->maxEntries,
                execution: $execution,
            ),
            budget: $budget,
            archiveSizeBytes: is_int($archiveSize) ? $archiveSize : null,
        );

        $dataEntry = GsfxCoreReader::findEntry($entries, 'data.xml');
        if (! $dataEntry instanceof ArchiveEntry || $dataEntry->isDirectory) {
            throw new GsfxUnreadableException('в контейнере отсутствует Data.xml');
        }

        $maxCoreBytes = TypedConfig::positiveInt('ai.prepare.gsfx_max_core_xml_mb', 16) * 1024 * 1024;
        if ($dataEntry->declaredSize > $maxCoreBytes) {
            throw new ArchiveValidationException('GSFX Data.xml превышает отдельный decoded-byte лимит', ArchiveViolation::ResourceLimit);
        }

        $workspace = PipelineTemporaryFile::createDirectory(prefix: 'gsfx_core_');

        try {
            $totalBytes = 0;
            $dataPath = $workspace.'/Data.xml';
            $this->extractor->extractEntry($localZip, 'zip', $dataEntry, $dataPath, $budget, $totalBytes, $deadlineAt);

            $propertiesPath = $workspace.'/Properties.txt';
            $propertiesEntry = GsfxCoreReader::findEntry($entries, 'properties.txt');
            if ($propertiesEntry instanceof ArchiveEntry && ! $propertiesEntry->isDirectory) {
                $this->extractor->extractEntry($localZip, 'zip', $propertiesEntry, $propertiesPath, $budget, $totalBytes, $deadlineAt);
            } else {
                file_put_contents($propertiesPath, '');
            }

            $outputPath = $workspace.'/parsed.json';
            $memoryLimit = config('ai.prepare.gsfx_parse_memory_limit', '256M');
            $timeout = TypedConfig::positiveInt('ai.prepare.gsfx_parse_timeout_seconds', 60);
            if (! is_string($memoryLimit) || $memoryLimit === '') {
                throw new \UnexpectedValueException('ai.prepare.gsfx_parse_memory_limit must be a non-empty string.');
            }

            $runner = new IsolatedPhpRunner($this->tools ?? new BoundedToolProcess);
            $deadline = Monotonic::seconds() + ArchiveWorkspaceHelper::boundedTimeout($timeout, $deadlineAt);
            $script = 'require $argv[1]; exit(\App\Services\Procurement\Prepare\Strategies\GsfxStrategy::runSubprocess($argv[2], $argv[3], $argv[4]));';

            try {
                $runner->run(
                    script: $script,
                    arguments: [$propertiesPath, $dataPath, $outputPath],
                    directory: $workspace,
                    deadline: $deadline,
                    memoryLimit: $memoryLimit,
                    execution: $execution,
                    phpBinary: TypedConfig::nonEmptyString('ai.tools.php_bin', PHP_BINARY),
                    reportStderr: true,
                );
            } catch (ToolCleanupUnconfirmed|ToolUnavailable $exception) {
                throw $exception;
            } catch (ToolFailed $exception) {
                throw new GsfxUnreadableException('изолированный GSFX parser завершился с ошибкой: '.$exception->getMessage(), previous: $exception);
            }

            if (! is_file($outputPath)) {
                throw new GsfxUnreadableException('изолированный GSFX parser не создал выходной файл.');
            }

            $payload = json_decode((string) file_get_contents($outputPath), true, flags: JSON_THROW_ON_ERROR);
            $dto = GsfxDocument::from($payload);
            $json = json_encode($dto, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
            $positions = $this->countGsfxPositions($dto->chapters);

            $gsfxWarnings = $this->collectGsfxWarnings($dto->chapters);
            $meta = [
                'tool' => 'gsfx-reader',
                'xml_inventory' => XmlInventory::read($dataPath),
                'gsfx_members' => OfficeObjects::gsfx($localZip),
                'program_version' => $dto->passport->program_version,
                'sections' => count($dto->chapters),
                'positions' => $positions,
                'unmapped' => $dto->unmapped,
            ];
            if ($gsfxWarnings !== []) {
                $meta['warnings'] = $gsfxWarnings;
            }

            return [
                'tool' => 'gsfx-reader',
                'kind' => RepresentationKind::StructuredXml,
                'json' => $json,
                'text' => $this->renderGsfxPreview($dto),
                'sections' => count($dto->chapters),
                'positions' => $positions,
                'meta' => $meta,
                'entries' => $entries,
                'budget' => $budget,
            ];
        } finally {
            PipelineTemporaryFile::deleteDirectory($workspace);
        }
    }

    /** @param list<GsfxChapter> $chapters */
    private function countGsfxPositions(array $chapters): int
    {
        $count = 0;
        foreach ($chapters as $chapter) {
            $count += count($chapter->positions) + $this->countGsfxPositions($chapter->chapters);
        }

        return $count;
    }

    /**
     * @param  list<GsfxChapter>  $chapters
     * @return list<string>
     */
    private function collectGsfxWarnings(array $chapters): array
    {
        $warnings = [];
        foreach ($chapters as $chapter) {
            foreach ($chapter->positions as $position) {
                foreach ($position->warnings as $warning) {
                    $warnings[$warning] = true;
                }
            }
            foreach ($this->collectGsfxWarnings($chapter->chapters) as $childWarning) {
                $warnings[$childWarning] = true;
            }
        }

        return array_keys($warnings);
    }

    private function renderGsfxPreview(GsfxDocument $doc): string
    {
        $lines = [
            trim(($doc->passport->object_name ?? '').' ('.($doc->passport->loc_num ?? '—').')'),
            'Нормативная база: '.($doc->passport->normative_base ?? '—'),
            'Метод расчёта: '.($doc->passport->calc_method ?? '—'),
            'Итого: '.($doc->passport->total ?? '—'),
            '',
        ];
        foreach ($doc->chapters as $chapter) {
            $this->appendGsfxChapterPreview($chapter, $lines, 2);
        }

        return implode("\n", $lines);
    }

    /** @param list<string> $lines */
    private function appendGsfxChapterPreview(GsfxChapter $chapter, array &$lines, int $level): void
    {
        $lines[] = str_repeat('#', min(6, $level)).' '.$chapter->caption;
        foreach ($chapter->positions as $pos) {
            $price = $pos->price_curr ?? $pos->price_base;
            $q = DecimalNormalizer::normalize($pos->quantity);
            $p = DecimalNormalizer::normalize($price);
            $total = ($q !== null && $p !== null) ? bcround(bcmul($q, $p, 3), 2) : '—';
            $lines[] = sprintf('%s. %s [%s] — %s %s x %s = %s', $pos->number ?? '—', $pos->name, $pos->code ?? '—', $pos->quantity ?? '—', $pos->unit ?? '', $price ?? '—', $total);
        }
        foreach ($chapter->chapters as $sub) {
            $this->appendGsfxChapterPreview($sub, $lines, $level + 1);
        }
    }

    /** @param array<string, mixed> $parsed */
    private function renderGgePreview(array $parsed): string
    {
        $lines = [
            'Схема ГГЭ: '.self::scalarString($parsed['schema_family'] ?? 'gge_unknown').' '.self::scalarString($parsed['schema_version'] ?? ''),
            'GUID: '.self::scalarString($parsed['guid'] ?? '—'),
            '',
        ];
        $items = is_array($parsed['items'] ?? null) ? $parsed['items'] : [];
        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }
            $lines[] = sprintf(
                '%s. %s [%s] — %s %s = %s',
                self::scalarString($item['num'] ?? '—'),
                self::scalarString($item['name'] ?? ''),
                self::scalarString($item['code'] ?? '—'),
                self::scalarString($item['quantity'] ?? '—'),
                self::scalarString($item['unit'] ?? ''),
                self::scalarString($item['price_cur'] ?? $item['price_base'] ?? '—'),
            );
        }

        return implode("\n", $lines);
    }

    /** @param array<string, mixed> $parsed */
    private function renderArpsPreview(array $parsed): string
    {
        $passport = is_array($parsed['passport'] ?? null) ? $parsed['passport'] : [];
        $lines = [
            'АРПС 1.10: '.self::scalarString($passport['doc_name'] ?? $passport['doc_num'] ?? '—'),
            'Итого: '.self::scalarString($passport['total_cost'] ?? '—'),
            '',
        ];
        $items = is_array($parsed['items'] ?? null) ? $parsed['items'] : [];
        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }
            $lines[] = sprintf(
                '%s. %s [%s] — %s %s = %s',
                self::scalarString($item['line_num'] ?? '—'),
                self::scalarString($item['name'] ?? ''),
                self::scalarString($item['code'] ?? '—'),
                self::scalarString($item['quantity'] ?? '—'),
                self::scalarString($item['unit'] ?? ''),
                self::scalarString($item['total_direct_cost'] ?? $item['direct_cost'] ?? '—'),
            );
        }

        return implode("\n", $lines);
    }

    private static function scalarString(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }
}

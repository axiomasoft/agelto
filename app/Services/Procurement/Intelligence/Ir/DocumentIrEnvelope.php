<?php

declare(strict_types=1);

namespace App\Services\Procurement\Intelligence\Ir;

use App\Enums\Procurement\Intelligence\Contract\PiiState;
use App\Services\Procurement\Prepare\DocxStructure;
use InvalidArgumentException;

/**
 * Версионированный канонический конверт `document-ir/1` (IR0.1, S12 §2/§3).
 *
 * Жёсткий инвариант 152-ФЗ: `piiState` никогда не может быть `PiiState::Unchecked` (0).
 */
final readonly class DocumentIrEnvelope
{
    public const string SCHEMA = 'document-ir/1';

    public const string BUILDER_VERSION = 'ir-builder/1.4';

    public const int KIND_FLOW = 1;

    public const int KIND_GRID = 2;

    public const int KIND_XML_TREE = 4;

    public const int KIND_LAYOUT = 8;

    public const int OCR_NATIVE = 1;

    public const int OCR_HIGH = 2;

    public const int OCR_LOW = 3;

    public const int STORAGE_INLINE_ZSTD = 1;

    public const int STORAGE_S3_BUNDLE = 2;

    public const int CODEC_ZSTD = 1;

    public const int CODEC_GZIP = 2;

    /**
     * @param  array<string, mixed>  $meta
     * @param  list<array<string, mixed>>  $outline
     * @param  list<array<string, mixed>>  $parts
     */
    public function __construct(
        public string $schema,
        public array $meta,
        public array $outline,
        public array $parts,
        public int $kindFlags,
        public int $ocrQuality,
        public PiiState $piiState,
        public int $redactorVersion,
        public string $structuralFingerprint,
        public string $builderVersion = self::BUILDER_VERSION,
        public ?string $sourceExt = null,
    ) {
        if ($schema !== self::SCHEMA) {
            throw new InvalidArgumentException("Неподдерживаемая схема IR: '{$schema}'. Ожидается '".self::SCHEMA."'.");
        }

        if ($piiState === PiiState::Unchecked) {
            throw new InvalidArgumentException('DocumentIrEnvelope запрещает pii_state=unchecked (0). Требуется clean (1) или redacted (2).');
        }

        if ($redactorVersion <= 0) {
            throw new InvalidArgumentException('redactorVersion должен быть положительным целым числом.');
        }

        if (! in_array($ocrQuality, [self::OCR_NATIVE, self::OCR_HIGH, self::OCR_LOW], true)) {
            throw new InvalidArgumentException("Недопустимый ocr_quality: {$ocrQuality}. Ожидается 1|2|3.");
        }

        if ($kindFlags < 0 || $kindFlags > 15) {
            throw new InvalidArgumentException("Недопустимый kind_flags: {$kindFlags}. Ожидается 0..15.");
        }

        if (preg_match('/^[0-9a-f]{64}$/D', strtolower($structuralFingerprint)) !== 1) {
            throw new InvalidArgumentException('structuralFingerprint должен быть 64-символьным SHA-256 hex.');
        }
    }

    /**
     * @return array{schema: string, meta: array<string, mixed>, outline: list<array<string, mixed>>, parts: list<array<string, mixed>>}
     */
    public function toArray(): array
    {
        return [
            'schema' => $this->schema,
            'meta' => $this->meta,
            'outline' => $this->outline,
            'parts' => $this->parts,
        ];
    }

    /**
     * Physical, one-based coordinates. Neither framing rows nor the leading
     * Excel row number are document cells. A flow row denotes a single block.
     *
     * @return iterable<int,array<int,string>>
     */
    public function sourceRows(int $partIndex): iterable
    {
        $part = $this->parts[$partIndex] ?? [];
        if (isset($part['word_rows_v2']) || isset($part['word_rows'])) {
            yield from DocxStructure::rows($part);
        } elseif (($part['kind'] ?? null) === 'flow' && is_array($part['blocks'] ?? null)) {
            foreach (array_values($part['blocks']) as $index => $block) {
                if (is_array($block) && is_string($block['text'] ?? null)) {
                    yield $index + 1 => [1 => $block['text']];
                }
            }
        } elseif (($part['kind'] ?? null) === 'grid' && isset($part['source_sheet'])) {
            yield from GridAddresses::rows($part);
        }
    }

    /**
     * Physical values on service and hidden sheets excluded from the display grid.
     * No synthetic rows are added to prepared bytes or billable positions.
     *
     * @return array<int,array<int,array<int,string>>>
     */
    public function supplementalRows(): array
    {
        $sheets = $this->meta['source_sheets'] ?? [];
        if (! is_array($sheets) || ! array_is_list($sheets)) {
            return [];
        }
        $out = [];
        foreach ($sheets as $offset => $sheet) {
            if (! is_array($sheet) || ($sheet['grid'] ?? null) !== null || ($sheet['truncated'] ?? null) !== false
                || ($sheet['observations_incomplete'] ?? null) !== false || ! is_array($sheet['extra'] ?? null)) {
                continue;
            }
            $rows = [];
            foreach ($sheet['extra'] as $entry) {
                if (! is_array($entry) || ! is_int($entry[0] ?? null) || ! is_int($entry[1] ?? null) || ! is_string($entry[2] ?? null)
                    || $entry[0] < 1 || $entry[1] < 1 || isset($rows[$entry[0]][$entry[1]])) {
                    continue 2;
                }
                $rows[$entry[0]][$entry[1]] = $entry[2];
            }
            if ($rows !== [] && count($rows) === ($sheet['row_count'] ?? null)) {
                ksort($rows);
                $out[$offset + 1] = $rows;
            }
        }

        return $out;
    }

    /** @return iterable<string,string> */
    public function sourceXml(): iterable
    {
        $events = $this->meta['xml_events'] ?? [];
        if (! is_array($events) || ! array_is_list($events)) {
            throw new InvalidArgumentException('Invalid XML events.');
        }
        $paths = [-1 => ''];
        foreach ($events as $index => $event) {
            if (! is_array($event) || ! is_int($event[0] ?? null) || ! isset($paths[$event[0]])) {
                throw new InvalidArgumentException('Invalid XML parent.');
            }
            $parent = $paths[$event[0]];
            if (count($event) === 2 && is_string($event[1])) {
                yield $parent => $event[1];

                continue;
            }
            if (! is_int($event[1] ?? null) || ! is_string($event[2] ?? null) || ! is_array($event[3] ?? null)) {
                throw new InvalidArgumentException('Invalid XML element.');
            }
            $path = $parent.'/'.$event[2].'['.$event[1].']';
            $paths[$index] = $path;
            foreach ($event[3] as $attr) {
                if (! is_array($attr) || ! is_string($attr[0] ?? null) || ! is_string($attr[1] ?? null)) {
                    throw new InvalidArgumentException('Invalid XML attribute.');
                }
                yield $path.'/@'.$attr[0] => $attr[1];
            }
        }
    }

    public function toCanonicalJson(): string
    {
        return json_encode(
            $this->toArray(),
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        );
    }

    public function toOutlineJson(): string
    {
        return json_encode(
            $this->outline,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        );
    }

    /**
     * @param  list<array<string, mixed>>  $parts
     */
    public static function computeKindFlags(array $parts): int
    {
        $flags = 0;
        foreach ($parts as $part) {
            $kind = $part['kind'] ?? null;
            $flags |= match ($kind) {
                'flow' => self::KIND_FLOW,
                'grid' => self::KIND_GRID,
                'xml_tree' => self::KIND_XML_TREE,
                'layout' => self::KIND_LAYOUT,
                default => 0,
            };
        }

        return $flags;
    }

    public static function ocrQualityCode(string|int|null $quality): int
    {
        if (is_int($quality)) {
            return in_array($quality, [self::OCR_NATIVE, self::OCR_HIGH, self::OCR_LOW], true)
                ? $quality
                : self::OCR_NATIVE;
        }

        return match (strtolower(trim((string) $quality))) {
            'ocr_high', 'high', '2' => self::OCR_HIGH,
            'ocr_low', 'low', '3' => self::OCR_LOW,
            default => self::OCR_NATIVE,
        };
    }

    public static function ocrQualityLabel(int $code): string
    {
        return match ($code) {
            self::OCR_HIGH => 'ocr_high',
            self::OCR_LOW => 'ocr_low',
            default => 'native',
        };
    }

    /**
     * @param  array<mixed>  $decoded
     */
    public static function fromDecoded(
        array $decoded,
        string $structuralFingerprint,
        PiiState $piiState,
        int $redactorVersion,
        int $kindFlags,
        int $ocrQuality,
        string $builderVersion,
        ?string $sourceExt,
    ): self {
        $schema = is_string($decoded['schema'] ?? null) ? $decoded['schema'] : '';
        /** @var array<string, mixed> $meta */
        $meta = is_array($decoded['meta'] ?? null) ? $decoded['meta'] : [];
        $rawOutline = is_array($decoded['outline'] ?? null) && array_is_list($decoded['outline']) ? $decoded['outline'] : [];
        $rawParts = is_array($decoded['parts'] ?? null) && array_is_list($decoded['parts']) ? $decoded['parts'] : [];

        /** @var list<array<string, mixed>> $outline */
        $outline = array_values(array_filter($rawOutline, static fn (mixed $item): bool => is_array($item)));
        /** @var list<array<string, mixed>> $parts */
        $parts = array_values(array_filter($rawParts, static fn (mixed $item): bool => is_array($item)));

        return new self(
            schema: $schema,
            meta: $meta,
            outline: $outline,
            parts: $parts,
            kindFlags: $kindFlags,
            ocrQuality: $ocrQuality,
            piiState: $piiState,
            redactorVersion: $redactorVersion,
            structuralFingerprint: strtolower($structuralFingerprint),
            builderVersion: $builderVersion,
            sourceExt: $sourceExt,
        );
    }
}

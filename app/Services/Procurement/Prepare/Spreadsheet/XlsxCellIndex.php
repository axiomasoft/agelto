<?php

declare(strict_types=1);

namespace App\Services\Procurement\Prepare\Spreadsheet;

use Closure;
use HashContext;
use UnexpectedValueException;

/**
 * Index literal physical cells independently of the display grid. Raw records
 * belong to the private source tier. Only counters and digests may enter IR.
 *
 * @phpstan-type Index array{schema:string,source:string,sheets:int,cells:int,formulas:int,bytes:int,digest:string,blocks:list<array{int,int,int,string}>}
 */
final class XlsxCellIndex
{
    private const BLOCK_BYTES = 262144;

    private const BLOCK_CELLS = 2048;

    private int $sheet = 0;

    private int $first = 0;

    private int $cells = 0;

    private int $formulas = 0;

    private int $bytes = 0;

    private int $count = 0;

    private string $buffer = '';

    private HashContext $hash;

    /** @var list<array{int,int,int,string}> */
    private array $blocks = [];

    /** @param (Closure(string):void)|null $sink */
    private function __construct(private readonly ?Closure $sink, private readonly ?XlsxCheckpoints $checkpoints)
    {
        $this->hash = hash_init('sha256');
    }

    /**
     * A sink may only stage blocks. Publish after validation of the complete stream.
     *
     * @param  (Closure(string):void)|null  $sink
     * @return Index
     */
    public static function build(string $path, ?Closure $sink = null, ?XlsxCheckpoints $checkpoints = null): array
    {
        if (str_contains($path, '://') || ! is_file($path) || filesize($path) > 67108864
            || ! is_string($sha = hash_file('sha256', $path))) {
            throw new UnexpectedValueException('Invalid cell source.');
        }
        if ($sink !== null && $checkpoints !== null) {
            throw new UnexpectedValueException('Incompatible cell destinations.');
        }
        $index = new self($sink, $checkpoints);
        RawSpreadsheetNumericReader::streamCells($path, $index);
        $index->flush();
        if ($index->sheet < 1 || hash_file('sha256', $path) !== $sha) {
            throw new UnexpectedValueException('Unstable cell source.');
        }

        return ['schema' => 'xlsx-cells/1', 'source' => $sha, 'sheets' => $index->sheet, 'cells' => $index->cells,
            'formulas' => $index->formulas, 'bytes' => $index->bytes, 'digest' => hash_final($index->hash), 'blocks' => $index->blocks];
    }

    /**
     * Resume a private consumer at the first uncommitted block. The caller
     * supplies an authorized version's hash and an immutable staged source.
     * A checkpoint is scoped to (source, index digest, consumer version).
     *
     * @param  Closure(int,string):void  $consume
     */
    public static function replay(string $path, string $source, mixed $index, int $next, Closure $consume): void
    {
        $plan = self::normalize($index);
        if ($plan === null || $plan['source'] !== $source || $next < 0 || $next > count($plan['blocks'])
            || str_contains($path, '://') || ! is_file($path) || filesize($path) > 67108864 || hash_file('sha256', $path) !== $source) {
            throw new UnexpectedValueException('Invalid cell checkpoint.');
        }
        $position = 0;
        $actual = self::build($path, static function (string $data) use (&$position, $plan, $next, $consume): void {
            $block = $plan['blocks'][$position] ?? null;
            if ($block === null || $block[3] !== hash('sha256', $data) || $block[2] !== strlen($data)
                || $block[1] !== substr_count($data, "\n") || ! str_starts_with($data, '['.$block[0].',')) {
                throw new UnexpectedValueException('Cell checkpoint mismatch.');
            }
            if ($position >= $next) {
                $consume($position, $data);
            }
            $position++;
        });
        if ($actual !== $plan) {
            throw new UnexpectedValueException('Incomplete cell replay.');
        }
    }

    /** @param array<string,mixed> $manifest */
    public static function attach(string $path, array &$manifest): void
    {
        $sheets = $manifest['source_sheets'] ?? null;
        if (! is_array($sheets) || ! array_any($sheets, static fn ($s): bool => is_array($s) && ($s['observations_incomplete'] ?? false) === true)) {
            return;
        }
        try {
            $manifest['cell_index'] = self::build($path);
        } catch (UnexpectedValueException) {
            // Do not clear observations_incomplete or allow source eviction.
            $manifest['cell_index_unavailable'] = true;
        }
    }

    /** @return Index|null */
    public static function normalize(mixed $data): ?array
    {
        if (! is_array($data) || ($data['schema'] ?? null) !== 'xlsx-cells/1'
            || ! self::digest($data['source'] ?? null) || ! self::digest($data['digest'] ?? null)
            || ! is_int($data['sheets'] ?? null) || $data['sheets'] < 1 || $data['sheets'] > 1024
            || ! is_array($data['blocks'] ?? null) || ! array_is_list($data['blocks']) || count($data['blocks']) > 4096) {
            return null;
        }
        $cells = $bytes = $last = 0;
        $blocks = [];
        foreach ($data['blocks'] as $block) {
            if (! is_array($block) || ! array_is_list($block) || count($block) !== 4
                || ! is_int($block[0]) || $block[0] < max(1, $last) || $block[0] > $data['sheets']
                || ! is_int($block[1]) || $block[1] < 1 || $block[1] > self::BLOCK_CELLS
                || ! is_int($block[2]) || $block[2] < 1 || $block[2] > self::BLOCK_BYTES
                || ! self::digest($block[3])) {
                return null;
            }
            $blocks[] = [$block[0], $block[1], $block[2], $block[3]];
            $last = $block[0];
            $cells += $block[1];
            $bytes += $block[2];
        }
        if (($data['cells'] ?? null) !== $cells || ($data['bytes'] ?? null) !== $bytes || $bytes > 134217728
            || ! is_int($data['formulas'] ?? null) || $data['formulas'] < 0 || $data['formulas'] > $cells) {
            return null;
        }

        return ['schema' => 'xlsx-cells/1', 'source' => $data['source'], 'sheets' => $data['sheets'], 'cells' => $cells,
            'formulas' => $data['formulas'], 'bytes' => $bytes, 'digest' => $data['digest'], 'blocks' => $blocks];
    }

    /** @phpstan-assert-if-true string $value */
    private static function digest(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[a-f0-9]{64}$/D', $value) === 1;
    }

    /** @internal */
    public function beginSheet(int $crc, int $size): bool
    {
        $this->sheet++;
        $this->first = count($this->blocks);
        $checkpoints = $this->checkpoints;
        if ($checkpoints === null || ($marker = $checkpoints->pending('sheet', $this->sheet)) === null) {
            return false;
        }
        $saved = json_decode($marker, true, 4, JSON_THROW_ON_ERROR);
        if (! is_array($saved) || ($saved['crc'] ?? null) !== $crc || ($saved['size'] ?? null) !== $size
            || ($saved['first'] ?? null) !== $this->first || ! is_int($saved['end'] ?? null)
            || $saved['end'] < $this->first || $saved['end'] > 4096 || ! is_int($saved['formulas'] ?? null)) {
            throw new UnexpectedValueException('Invalid sheet checkpoint.');
        }
        for ($n = $this->first; $n < $saved['end']; $n++) {
            $data = $checkpoints->pending('cells', $n);
            if ($data === null || ! str_starts_with($data, '['.$this->sheet.',')
                || ($count = substr_count($data, "\n")) < 1 || $count > self::BLOCK_CELLS
                || ($this->bytes += strlen($data)) > 134217728) {
                throw new UnexpectedValueException('Incomplete sheet checkpoint.');
            }
            $this->cells += $count;
            hash_update($this->hash, $data);
            $this->blocks[] = [$this->sheet, $count, strlen($data), hash('sha256', $data)];
        }
        if ($saved['formulas'] < $this->formulas || $saved['formulas'] > $this->cells
            || ($saved['digest'] ?? null) !== hash_final(hash_copy($this->hash))) {
            throw new UnexpectedValueException('Sheet checkpoint mismatch.');
        }
        $this->formulas = $saved['formulas'];

        return true;
    }

    /** @internal */
    public function endSheet(int $crc, int $size): void
    {
        $this->flush();
        $this->checkpoints?->stage('sheet', $this->sheet, json_encode([
            'crc' => $crc, 'size' => $size, 'first' => $this->first, 'end' => count($this->blocks),
            'formulas' => $this->formulas, 'digest' => hash_final(hash_copy($this->hash)),
        ], JSON_THROW_ON_ERROR));
    }

    /** @internal
     * @param  list<string|null>  $cell
     */
    public function append(array $cell): void
    {
        $cell[0] = $this->sheet;
        $line = json_encode($cell, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_LINE_TERMINATORS)."\n";
        $length = strlen($line);
        $this->bytes += $length;
        if ($length > self::BLOCK_BYTES || $this->bytes > 134217728) {
            throw new UnexpectedValueException('Cell stream limit.');
        }
        if ($this->count === self::BLOCK_CELLS || strlen($this->buffer) + $length > self::BLOCK_BYTES) {
            $this->flush();
        }
        $this->count++;
        $this->cells++;
        $this->formulas += (int) (($cell[4] ?? null) !== null);
        $this->buffer .= $line;
    }

    private function flush(): void
    {
        if ($this->buffer === '') {
            return;
        }
        if (count($this->blocks) >= 4096) {
            throw new UnexpectedValueException('Too many cell blocks.');
        }
        hash_update($this->hash, $this->buffer);
        $this->blocks[] = [$this->sheet, $this->count, strlen($this->buffer), hash('sha256', $this->buffer)];
        $this->checkpoints?->stage('cells', count($this->blocks) - 1, $this->buffer);
        if ($this->sink !== null) {
            ($this->sink)($this->buffer);
        }
        $this->buffer = '';
        $this->count = 0;
    }

    /** @param resource $stream
     * @return \Generator<int,string>
     */
    public static function restore($stream, mixed $index, string $source): \Generator
    {
        $plan = self::normalize($index);
        if ($plan === null || $plan['source'] !== $source) {
            throw new UnexpectedValueException('Wrong cell index.');
        }
        $hash = hash_init('sha256');
        foreach ($plan['blocks'] as $block) {
            $header = fread($stream, 4);
            $size = is_string($header) && strlen($header) === 4 ? (unpack('Nsize', $header)['size'] ?? 0) : 0;
            if (! is_int($size) || $size < 1 || $size > self::BLOCK_BYTES + 1024) {
                throw new UnexpectedValueException('Invalid frame length.');
            }
            $compressed = stream_get_contents($stream, $size);
            $raw = is_string($compressed) && strlen($compressed) === $size ? @gzdecode($compressed, $block[2]) : false;
            if (! is_string($raw) || strlen($raw) !== $block[2] || hash('sha256', $raw) !== $block[3]
                || substr_count($raw, "\n") !== $block[1]) {
                throw new UnexpectedValueException('Corrupt cell frame.');
            }
            hash_update($hash, $raw);
            yield $raw;
        }
        if (fread($stream, 1) !== '' || hash_final($hash) !== $plan['digest']) {
            throw new UnexpectedValueException('Cell stream mismatch.');
        }
    }

    /** @param resource $stream */
    public static function write($stream, string $block): void
    {
        $compressed = gzencode($block, 4);
        if ($compressed === false || fwrite($stream, pack('N', strlen($compressed)).$compressed) !== strlen($compressed) + 4) {
            throw new UnexpectedValueException('Cell frame write failed.');
        }
    }
}

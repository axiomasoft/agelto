<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Intelligence\Ir;

use App\Services\Procurement\Intelligence\Ir\DocumentIrEnvelope;
use App\Services\Procurement\Prepare\Spreadsheet\XlsxCellIndex;
use App\Services\Procurement\Prepare\Spreadsheet\XlsxXmlParts;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Private source tier, never an input to search or a prompt. Authorize
 * through CurrentDocumentIr. Authenticated bindings prevent moving a
 * ciphertext between parts, versions of the envelope or source hashes.
 *
 * @phpstan-import-type Index from XlsxCellIndex
 * @phpstan-import-type Part from XlsxXmlParts
 *
 * @phpstan-type Directory array{index:Index,parts:list<Part>}
 */
final readonly class WorkbookBlocks
{
    private const TABLE = 'intel_workbook_blocks';

    public function __construct(private string $sha, private string $irHash) {}

    public static function forEnvelope(string $sha, DocumentIrEnvelope $ir): self
    {
        return new self($sha, hash('sha256', $ir->toCanonicalJson()));
    }

    /** No network or object store access under this lock. A crash rolls back the entire replacement. */
    public function persist(string $path, mixed $expected): void
    {
        $db = DB::connection('intel');
        $db->transaction(function () use ($db, $path, $expected): void {
            $parent = $db->table('intel_document_ir')->where('content_sha256', $this->sha)
                ->where('ir_sha256', $this->irHash)->whereNull('redacted_at')->lockForUpdate()->first(['ir_sha256']);
            if (! $parent) {
                throw new RuntimeException('Stale workbook snapshot.');
            }
            $db->table(self::TABLE)->where('content_sha256', $this->sha)->delete();
            $number = 0;
            $index = XlsxCellIndex::build($path, function (string $data) use (&$number): void {
                $this->write('cells', $number++, $data);
            });
            if ($index['source'] !== $this->sha || ($expected !== null && $expected !== $index)) {
                throw new RuntimeException('Workbook index conflict.');
            }
            $parts = XlsxXmlParts::capture($path, $this->sha, function (int $n, string $data): void {
                $this->write('xml', $n, $data);
            });
            $this->write('directory', 0, json_encode(compact('index', 'parts'), JSON_THROW_ON_ERROR));
        });
    }

    public function assertActive(): void
    {
        if (! DB::connection('intel')->table('intel_document_ir')->useWritePdo()
            ->where('content_sha256', $this->sha)->where('ir_sha256', $this->irHash)->whereNull('redacted_at')->exists()) {
            throw new RuntimeException('Stale workbook snapshot.');
        }
    }

    /** @return Directory */
    public function directory(): array
    {
        /** @var Directory $directory */
        $directory = json_decode($this->read('directory', 0), true, 12, JSON_THROW_ON_ERROR);
        if (XlsxCellIndex::normalize($directory['index']) !== $directory['index'] || $directory['index']['source'] !== $this->sha) {
            throw new RuntimeException('Invalid private workbook index.');
        }

        return $directory;
    }

    /** @param array{int,int,int,string} $block */
    public function cells(int $number, array $block): string
    {
        $data = $this->read('cells', $number);
        if (strlen($data) !== $block[2] || hash('sha256', $data) !== $block[3]) {
            throw new RuntimeException('Invalid workbook block.');
        }

        return $data;
    }

    /**
     * @param  Part  $part
     * @return \Generator<int,string>
     */
    public function xml(array $part): \Generator
    {
        $hash = hash_init('sha256');
        $size = 0;
        for ($n = 0; $n < $part['count']; $n++) {
            $chunk = $this->read('xml', $part['first'] + $n);
            hash_update($hash, $chunk);
            $size += strlen($chunk);
            yield $chunk;
        }
        if ($size !== $part['size'] || hash_final($hash) !== $part['sha256']) {
            throw new RuntimeException('Incomplete XML part.');
        }
    }

    private function binding(string $stream, int $number): string
    {
        return "xlsx-private/1:{$this->sha}:{$this->irHash}:$stream:$number:";
    }

    private function write(string $stream, int $number, string $data): void
    {
        $packed = gzencode($data, 4);
        if (strlen($data) > XlsxXmlParts::CHUNK || $packed === false) {
            throw new RuntimeException('Workbook block limit.');
        }
        DB::connection('intel')->table(self::TABLE)->insert([
            'content_sha256' => $this->sha, 'stream' => $stream, 'ordinal' => $number,
            'ciphertext' => Crypt::encryptString($this->binding($stream, $number).$packed),
        ]);
        if ($this->read($stream, $number) !== $data) {
            throw new RuntimeException('Workbook readback failed.');
        }
    }

    private function read(string $stream, int $number): string
    {
        $cipher = DB::connection('intel')->table(self::TABLE.' as b')->useWritePdo()
            ->join('intel_document_ir as ir', 'ir.content_sha256', '=', 'b.content_sha256')
            ->where('b.content_sha256', $this->sha)->where('ir.ir_sha256', $this->irHash)->whereNull('ir.redacted_at')
            ->where('b.stream', $stream)->where('b.ordinal', $number)->value('b.ciphertext');
        if (! is_string($cipher)) {
            throw new RuntimeException('Workbook block unavailable.');
        }
        $prefix = $this->binding($stream, $number);
        $raw = Crypt::decryptString($cipher);
        if (! str_starts_with($raw, $prefix) || ! is_string($bytes = gzdecode(substr($raw, strlen($prefix)), XlsxXmlParts::CHUNK))) {
            throw new RuntimeException('Workbook block binding failed.');
        }

        return $bytes;
    }
}

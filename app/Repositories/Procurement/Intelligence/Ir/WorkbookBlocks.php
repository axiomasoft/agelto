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

    /**
     * Commit each block separately. A fresh process may resume only the identical source.
     * Set restart to discard a damaged *pending* copy and rebuild behind the active one.
     *
     * @param  (\Closure(string,int):void)|null  $committed
     */
    public function persist(string $path, mixed $expected, ?\Closure $committed = null, bool $restart = false): void
    {
        $db = DB::connection('intel');
        if ($db->transactionLevel() !== 0 || str_contains($path, '://') || ! is_file($path)
            || filesize($path) > 67108864 || hash_file('sha256', $path) !== $this->sha) {
            throw new RuntimeException('Workbook source mismatch.');
        }
        if ($expected !== null && (XlsxCellIndex::normalize($expected) !== $expected || $expected['source'] !== $this->sha)) {
            throw new RuntimeException('Workbook index conflict.');
        }
        $key = ['xlsx-private/1:'.$this->sha];
        if ($db->scalar('SELECT pg_try_advisory_lock(hashtextextended(?,0))', $key, false) !== true) {
            throw new RuntimeException('Workbook write already in progress.');
        }
        try {
            $this->assertActive();
            $write = new WorkbookWrite($this->sha, $this->irHash, $this->encrypt(...), $this->decrypt(...), $committed);
            if ($restart) {
                $write->discard();
            } elseif (! $write->hasPending() && $db->table(self::TABLE)->useWritePdo()->where('content_sha256', $this->sha)->where('stream', 'directory')->exists()) {
                $directory = $this->directory();
                if ($expected !== null && $expected !== $directory['index']) {
                    throw new RuntimeException('Workbook index conflict.');
                }
                foreach ($directory['index']['blocks'] as $n => $block) {
                    $this->cells($n, $block);
                }
                foreach ($directory['parts'] as $part) {
                    foreach ($this->xml($part) as $_) {
                        // Drain all authenticated XML chunks through the final hash check.
                    }
                }

                return;
            }
            $index = XlsxCellIndex::build($path, checkpoints: $write);
            if ($index['source'] !== $this->sha || ($expected !== null && $expected !== $index)) {
                throw new RuntimeException('Workbook index conflict.');
            }
            $parts = XlsxXmlParts::capture($path, $this->sha, $write);
            $directory = json_encode(compact('index', 'parts'), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            if (strlen($directory) > XlsxXmlParts::CHUNK) {
                $chunks = str_split($directory, XlsxXmlParts::CHUNK);
                if (count($chunks) > 16) {
                    throw new RuntimeException('Workbook directory limit.');
                }
                foreach ($chunks as $n => $chunk) {
                    $write->stage('directory', $n + 1, $chunk);
                }
                $directory = json_encode(['chunks' => count($chunks), 'sha256' => hash('sha256', $directory)], JSON_THROW_ON_ERROR);
            }
            $write->stage('directory', 0, $directory);
            if (hash_file('sha256', $path) !== $this->sha) {
                throw new RuntimeException('Workbook source mismatch.');
            }
            $write->publish();
        } finally {
            $db->scalar('SELECT pg_advisory_unlock(hashtextextended(?,0))', $key, false);
        }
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
        $directory = json_decode($this->read('directory', 0), true, 12, JSON_THROW_ON_ERROR);
        if (is_array($directory) && isset($directory['chunks'])) {
            if (! is_int($directory['chunks']) || $directory['chunks'] < 2 || $directory['chunks'] > 16) {
                throw new RuntimeException('Workbook directory limit.');
            }
            $json = '';
            for ($n = 1; $n <= $directory['chunks']; $n++) {
                $json .= $this->read('directory', $n);
            }
            if (hash('sha256', $json) !== ($directory['sha256'] ?? null)) {
                throw new RuntimeException('Workbook directory mismatch.');
            }
            $directory = json_decode($json, true, 12, JSON_THROW_ON_ERROR);
        }
        /** @var Directory $directory */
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

    private function encrypt(string $stream, int $number, string $data): string
    {
        $packed = gzencode($data, 4);
        if (strlen($data) > XlsxXmlParts::CHUNK || $packed === false) {
            throw new RuntimeException('Workbook block limit.');
        }

        return Crypt::encryptString($this->binding($stream, $number).$packed);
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

        return $this->decrypt($stream, $number, $cipher);
    }

    private function decrypt(string $stream, int $number, string $cipher): string
    {
        $prefix = $this->binding($stream, $number);
        $raw = Crypt::decryptString($cipher);
        if (! str_starts_with($raw, $prefix) || ! is_string($bytes = gzdecode(substr($raw, strlen($prefix)), XlsxXmlParts::CHUNK))) {
            throw new RuntimeException('Workbook block binding failed.');
        }

        return $bytes;
    }
}

<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Intelligence\Ir;

use App\Services\Procurement\Prepare\Spreadsheet\XlsxCheckpoints;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** @internal Staging is never a source for readers. Only the final transaction changes published blocks. */
final class WorkbookWrite implements XlsxCheckpoints
{
    private const TABLE = 'intel_workbook_staging';

    /** @var array<string,string> */
    private array $checked = [];

    /**
     * @param  Closure(string,int,string):string  $encrypt
     * @param  Closure(string,int,string):string  $decrypt
     * @param  (Closure(string,int):void)|null  $committed
     */
    public function __construct(
        private readonly string $sha,
        private readonly string $irHash,
        private readonly Closure $encrypt,
        private readonly Closure $decrypt,
        private readonly ?Closure $committed,
    ) {}

    public function hasPending(): bool
    {
        return $this->rows()->exists();
    }

    public function pending(string $stream, int $ordinal): ?string
    {
        $cipher = $this->rows()->where('stream', $stream)->where('ordinal', $ordinal)->value('ciphertext');
        if (! is_string($cipher)) {
            return null;
        }
        $plain = ($this->decrypt)($stream, $ordinal, $cipher);
        $this->checked["$stream:$ordinal"] = hash('sha256', $cipher);

        return $plain;
    }

    public function stage(string $stream, int $ordinal, string $bytes): void
    {
        $previous = $this->pending($stream, $ordinal);
        if ($previous !== null) {
            if ($previous !== $bytes) {
                throw new RuntimeException('Workbook checkpoint conflict.');
            }

            return;
        }
        $ciphertext = ($this->encrypt)($stream, $ordinal, $bytes);
        DB::connection('intel')->transaction(function () use ($stream, $ordinal, $ciphertext, $bytes): void {
            $this->lockSource();
            $this->rows()->insert(['content_sha256' => $this->sha, 'stream' => $stream, 'ordinal' => $ordinal, 'ciphertext' => $ciphertext]);
            if ($this->pending($stream, $ordinal) !== $bytes) {
                throw new RuntimeException('Workbook readback failed.');
            }
        });
        if ($this->committed !== null) {
            ($this->committed)($stream, $ordinal);
        }
    }

    /** A corrupt unfinished copy may be discarded without touching the last published directory. */
    public function discard(): void
    {
        DB::connection('intel')->transaction(function (): void {
            $this->lockSource();
            $this->rows()->delete();
        });
    }

    public function publish(): void
    {
        $db = DB::connection('intel');
        $db->transaction(function () use ($db): void {
            $this->lockSource();
            // Detect loss or corruption *after* readback. Do not copy ciphertext into PHP at publication.
            $actual = $this->rows()->lockForUpdate()->selectRaw(
                "stream || ':' || ordinal AS address, encode(sha256(convert_to(ciphertext,'UTF8')),'hex') AS digest",
            )->pluck('digest', 'address')->all();
            ksort($actual);
            ksort($this->checked);
            if (! isset($this->checked['directory:0']) || $actual !== $this->checked) {
                throw new RuntimeException('Workbook staging changed.');
            }
            $columns = ['content_sha256', 'stream', 'ordinal', 'ciphertext'];
            $active = $db->table('intel_workbook_blocks');
            $active->where('content_sha256', $this->sha)->delete();
            $active->insertUsing($columns, $this->rows()->select($columns)->whereIn('stream', ['cells', 'xml', 'directory']));
            $this->rows()->delete();
        });
    }

    private function rows(): Builder
    {
        return DB::connection('intel')->table(self::TABLE)->useWritePdo()->where('content_sha256', $this->sha);
    }

    private function lockSource(): void
    {
        $parent = DB::connection('intel')->table('intel_document_ir')->where('content_sha256', $this->sha)
            ->where('ir_sha256', $this->irHash)->whereNull('redacted_at')->lockForUpdate()->first(['ir_sha256']);
        if (! $parent) {
            throw new RuntimeException('Stale workbook snapshot.');
        }
    }
}

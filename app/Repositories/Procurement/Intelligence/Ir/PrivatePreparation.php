<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Intelligence\Ir;

use App\Enums\Procurement\Document\RepresentationKind;
use App\Enums\Procurement\Intelligence\Contract\PiiState;
use App\Services\Procurement\Intelligence\Ir\DocumentIrEnvelope;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Private source data only. Call after version and access checks. Never pass
 * to public IR, model inputs, search, retention proof or application logs.
 */
final readonly class PrivatePreparation
{
    private const TABLE = 'intel_private_preparations';

    private const CHUNK = 262144;

    private function __construct(private string $sha, private string $digest, private string $prepared) {}

    public static function forEnvelope(string $sha, DocumentIrEnvelope $ir): ?self
    {
        if (! config()->boolean('intel.ir.enabled') || ! config()->boolean('intel.ir.private_preparations')
            || ! preg_match('/^[a-f0-9]{64}$/D', $sha)
            || $ir->piiState === PiiState::Unchecked
            || ($ir->piiState !== PiiState::Redacted && $ir->ocrQuality !== DocumentIrEnvelope::OCR_LOW)
            || ! in_array($ir->meta['representation'] ?? null, [RepresentationKind::TextGrid->value, RepresentationKind::Text->value, RepresentationKind::PdfOcr->value], true)) {
            return null;
        }
        $hash = $ir->meta['prepared_sha256'] ?? null;

        return is_string($hash) && preg_match('/^[a-f0-9]{64}$/D', $hash)
            ? new self($sha, hash('sha256', $ir->toCanonicalJson()), $hash) : null;
    }

    private function binding(int $index): string
    {
        return "private-prepared/1:{$this->sha}:{$this->digest}:{$this->prepared}:$index:";
    }

    /** @phpstan-impure Recheck for a committed withdrawal after reading the blocks. */
    private function active(bool $lock = false): bool
    {
        $query = DB::connection('intel')->table('intel_document_ir')->useWritePdo()
            ->where('content_sha256', $this->sha)->whereNull('redacted_at');
        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->value('ir_sha256') === $this->digest;
    }

    public function persist(#[\SensitiveParameter] string $bytes): void
    {
        if ($bytes === '' || strlen($bytes) > 32 * self::CHUNK || hash('sha256', $bytes) !== $this->prepared) {
            throw new RuntimeException('Invalid private preparation.');
        }
        $db = DB::connection('intel');
        $db->transaction(function () use ($db, $bytes): void {
            if (! $this->active(true)) {
                throw new RuntimeException('Private preparation unavailable.');
            }
            $rows = $db->table(self::TABLE)->where('content_sha256', $this->sha);
            if (! $rows->exists()) {
                for ($i = 0; $i * self::CHUNK < strlen($bytes); $i++) {
                    $packed = gzencode(substr($bytes, $i * self::CHUNK, self::CHUNK), 4);
                    if (! is_string($packed)) {
                        throw new RuntimeException('Private preparation compression failed.');
                    }
                    $db->table(self::TABLE)->insert(['content_sha256' => $this->sha, 'ordinal' => $i,
                        'ciphertext' => Crypt::encryptString($this->binding($i).$packed)]);
                }
            }
            if ($this->read() !== $bytes) {
                throw new RuntimeException('Private preparation readback failed.');
            }
        });
    }

    public function read(): ?string
    {
        if (! config()->boolean('intel.ir.enabled') || ! config()->boolean('intel.ir.private_preparations') || ! $this->active()) {
            return null;
        }
        $rows = DB::connection('intel')->table(self::TABLE)->useWritePdo()
            ->where('content_sha256', $this->sha)->orderBy('ordinal')->get(['ordinal', 'ciphertext']);
        $bytes = '';
        foreach ($rows as $i => $row) {
            $prefix = $this->binding($i);
            if (! is_string($row->ciphertext) || $row->ordinal !== $i || strlen($bytes) !== self::CHUNK * $i) {
                throw new RuntimeException('Invalid private preparation order.');
            }
            $decoded = Crypt::decryptString($row->ciphertext);
            if (! str_starts_with($decoded, $prefix)
                || ! is_string($chunk = gzdecode(substr($decoded, strlen($prefix)), self::CHUNK)) || $chunk === '') {
                throw new RuntimeException('Invalid private preparation block.');
            }
            $bytes .= $chunk;
        }

        return $bytes !== '' && hash('sha256', $bytes) === $this->prepared && $this->active() ? $bytes : null;
    }
}

<?php

declare(strict_types=1);

namespace App\Services\Procurement\Intelligence\Ir;

use App\Repositories\Procurement\Ai\PipelineRunStateRepository;
use App\Services\Procurement\Process\Infrastructure\ProcessLog;
use App\Support\Database\TransactionGuard;
use RuntimeException;
use Throwable;

/** An IR receipt proves a specific prepared input can be reproduced. It never certifies the analysis. */
final readonly class DocumentIrProof
{
    public const string KEY = 'document_ir_receipt';

    public function __construct(private DocumentIrStore $store, private PipelineRunStateRepository $states) {}

    public function publish(int $version, string $sha, string $preparedHash, DocumentIrEnvelope $ir): bool
    {
        TransactionGuard::forbidActive('Document IR verification');
        if (! $this->store->isEnabled()) {
            return false;
        }
        $this->store->put($sha, $ir);

        return $this->verifyExisting($version, $sha, $preparedHash, $ir);
    }

    public function verifyExisting(int $version, string $sha, string $preparedHash, ?DocumentIrEnvelope $expected = null): bool
    {
        TransactionGuard::forbidActive('Document IR verification');
        if (! $this->store->isEnabled()) {
            return false;
        }
        $read = $this->store->get($sha);
        if ($read === null || ($expected !== null && ($read != $expected || $read->toCanonicalJson() !== $expected->toCanonicalJson()))) {
            throw new RuntimeException('IR revoked or builder/content conflict.');
        }

        $exact = PreparedIrBytes::restore($read, $preparedHash) !== null;
        // A late reuse request for a different preparation cannot invalidate a good receipt.
        if (! $exact && $expected === null) {
            return false;
        }
        $this->states->putDocumentVersionState($version, self::KEY,
            json_encode($this->receipt($read, $sha, $preparedHash, $exact), JSON_THROW_ON_ERROR), ttlDays: null);

        return $exact;
    }

    public function recover(int $version, string $sha, string $preparedHash): ?string
    {
        $ir = $this->verifiedEnvelope($version, $sha, $preparedHash);

        return $ir === null ? null : PreparedIrBytes::restore($ir, $preparedHash);
    }

    public function verifiedEnvelope(int $version, string $sha, ?string $preparedHash = null): ?DocumentIrEnvelope
    {
        if (! $this->store->isEnabled()) {
            return null;
        }
        try {
            TransactionGuard::forbidActive('Document IR recovery');
            $json = $this->states->getDocumentVersionState($version, self::KEY, permanentOnly: true);
            if ($json === null) {
                return null;
            }
            $proof = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
            $ir = $this->store->get($sha);
            if ($ir === null || ! is_array($proof)) {
                return null;
            }
            $preparedHash ??= $ir->meta['prepared_sha256'] ?? null;
            if (! is_string($preparedHash)) {
                return null;
            }
            $expected = $this->receipt($ir, $sha, $preparedHash, true);
            ksort($expected);
            ksort($proof);
            if ($proof !== $expected) {
                return null;
            }

            return $ir;
        } catch (Throwable $failure) {
            ProcessLog::sinkFailed('document_ir_recovery', $failure);

            return null;
        }
    }

    /** @return array<string,int|string|bool> */
    private function receipt(DocumentIrEnvelope $ir, string $sha, string $preparedHash, bool $exact): array
    {
        return [
            'source' => $sha, 'prepared' => $preparedHash, 'builder' => $ir->builderVersion,
            'digest' => hash('sha256', $ir->toCanonicalJson()), 'parts' => count($ir->parts),
            'quality' => $ir->ocrQuality, 'exact' => $exact,
            ...($ir->builderVersion === DocumentIrEnvelope::BUILDER_VERSION
                ? ['structure_checked' => $exact && ($ir->meta['gaps'] ?? null) === []]
                : []),
        ];
    }
}

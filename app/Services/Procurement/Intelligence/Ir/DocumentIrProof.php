<?php

declare(strict_types=1);

namespace App\Services\Procurement\Intelligence\Ir;

use App\Repositories\Procurement\Intelligence\Ir\DocumentIrIssues;
use App\Repositories\Procurement\Intelligence\Ir\IrReceiptRepository;
use App\Repositories\Procurement\Intelligence\Ir\PrivatePreparation;
use App\Repositories\Procurement\Intelligence\Regions\RegionPlanRepository;
use App\Services\Procurement\Process\Infrastructure\ProcessLog;
use App\Support\Database\TransactionGuard;
use RuntimeException;
use Throwable;

/** An IR receipt proves a specific prepared input can be reproduced. It never certifies the analysis. */
final readonly class DocumentIrProof
{
    public const string KEY = 'document_ir_receipt';

    public function __construct(private DocumentIrStore $store, private IrReceiptRepository $receipts) {}

    public function publish(int $version, string $sha, string $preparedHash, DocumentIrEnvelope $ir, #[\SensitiveParameter] ?string $privateBytes = null): bool
    {
        TransactionGuard::forbidActive('Document IR verification');
        if (! $this->store->isEnabled() || ! $this->receipts->matches($version, $sha)) {
            return false;
        }
        if (($ir->meta['prepared_sha256'] ?? $preparedHash) !== $preparedHash) {
            throw new RuntimeException('Prepared IR input mismatch.');
        }
        $this->store->put($sha, $ir);

        $exact = $this->verifyExisting($version, $sha, $preparedHash, $ir);
        if (! $exact && $privateBytes !== null && ($storage = PrivatePreparation::forEnvelope($sha, $ir)) !== null
            && app(CurrentDocumentIr::class)->read($version, $sha) == $ir) {
            $storage->persist($privateBytes);
        }

        return $exact;
    }

    public function verifyExisting(int $version, string $sha, string $preparedHash, ?DocumentIrEnvelope $expected = null): bool
    {
        TransactionGuard::forbidActive('Document IR verification');
        if (! $this->store->isEnabled() || ! $this->receipts->matches($version, $sha)) {
            return false;
        }
        $read = $this->store->get($sha);
        if ($read === null || ($expected !== null && ($read != $expected || $read->toCanonicalJson() !== $expected->toCanonicalJson()))) {
            throw new RuntimeException('IR revoked or builder/content conflict.');
        }

        if (($read->meta['representation'] ?? null) === ZipDocumentIr::REPRESENTATION) {
            ZipDocumentIr::inventory($read);
            if (($read->meta['prepared_sha256'] ?? null) === $preparedHash) {
                $this->receipts->put($version, $this->receipt($version, $read, $sha, $preparedHash, false));
                DocumentIrIssues::directoryVerified($version);
            }

            // This verifies a directory, never a text representation or the original archive.
            return false;
        }

        $exact = PreparedIrBytes::restore($read, $preparedHash) !== null;
        // A late reuse request for a different preparation cannot invalidate a good receipt.
        // A partial snapshot is still useful when its input hash matches.
        if (! $exact && ($read->meta['prepared_sha256'] ?? null) !== $preparedHash) {
            return false;
        }
        // Keep the receipt as the final visibility marker. If planning fails,
        // reconcile can still find the version and repeat the idempotent writes.
        if (config()->boolean('intel.ir.region_dispatch')) {
            app(RegionPlanRepository::class)->record($version, $preparedHash, $read);
        }

        DocumentIrIssues::snapshot($version, $read, $exact);
        $this->receipts->put($version, $this->receipt($version, $read, $sha, $preparedHash, $exact));

        return $exact;
    }

    public function recover(int $version, string $sha, string $preparedHash): ?string
    {
        $ir = $this->verifiedEnvelope($version, $sha, $preparedHash);

        return $ir === null ? null : PreparedIrBytes::restore($ir, $preparedHash);
    }

    public function verifiedEnvelope(int $version, string $sha, ?string $preparedHash = null): ?DocumentIrEnvelope
    {
        return $this->readableEnvelope($version, $sha, $preparedHash, requireExact: true);
    }

    /** A verified partial snapshot may be inspected, never used as evidence for eviction. */
    public function readableEnvelope(int $version, string $sha, ?string $preparedHash = null, bool $requireExact = false): ?DocumentIrEnvelope
    {
        if (! $this->store->isEnabled()) {
            return null;
        }
        try {
            TransactionGuard::forbidActive('Document IR recovery');
            $json = $this->receipts->get($version, $sha);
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
            $exact = ($proof['exact'] ?? false) === true;
            if (! $exact && ($requireExact || ($ir->meta['prepared_sha256'] ?? null) !== $preparedHash)) {
                return null;
            }
            $expected = $this->receipt($version, $ir, $sha, $preparedHash, $exact);
            ksort($expected);
            ksort($proof);
            if ($proof !== $expected || ($exact && PreparedIrBytes::restore($ir, $preparedHash) === null)) {
                return null;
            }
            if (($ir->meta['representation'] ?? null) === ZipDocumentIr::REPRESENTATION) {
                ZipDocumentIr::inventory($ir);
            }

            return $ir;
        } catch (Throwable $failure) {
            ProcessLog::sinkFailed('document_ir_recovery', $failure);

            return null;
        }
    }

    /** @return array<string,int|string|bool> */
    private function receipt(int $version, DocumentIrEnvelope $ir, string $sha, string $preparedHash, bool $exact): array
    {
        return [
            ...(($ir->meta['representation'] ?? null) === ZipDocumentIr::REPRESENTATION
                ? ['directory_verified' => true, 'directory_complete' => ($ir->meta['coverage'] ?? null) === 'complete'] : []),
            ...($ir->builderVersion === DocumentIrEnvelope::BUILDER_VERSION ? ['version' => $version] : []),
            'source' => $sha, 'prepared' => $preparedHash, 'builder' => $ir->builderVersion,
            'digest' => hash('sha256', $ir->toCanonicalJson()), 'parts' => count($ir->parts),
            'quality' => $ir->ocrQuality, 'exact' => $exact,
            ...(in_array($ir->builderVersion, [DocumentIrEnvelope::BUILDER_VERSION, 'ir-builder/1.3'], true) ? ['schema' => $ir->schema] : []),
            ...(in_array($ir->builderVersion, [DocumentIrEnvelope::BUILDER_VERSION, 'ir-builder/1.3', 'ir-builder/1.2'], true)
                ? ['structure_checked' => $exact && ($ir->meta['gaps'] ?? null) === []]
                : []),
        ];
    }
}

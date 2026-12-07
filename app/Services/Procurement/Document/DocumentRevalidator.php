<?php

declare(strict_types=1);

namespace App\Services\Procurement\Document;

use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Repositories\Procurement\Document\DocumentWorkRepository;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use League\Flysystem\FilesystemException;

/** Allocates durable due cycles only. DocumentFeeder owns activation. */
final readonly class DocumentRevalidator
{
    public function __construct(private ProcessTransaction $transactions, private DocumentWorkRepository $works) {}

    public function recoverPreparationSources(): void
    {
        foreach ($this->works->preparationStorageWaits() as $work) {
            try {
                $present = Storage::disk($work->string('disk'))->fileExists($work->string('object_key'));
            } catch (FilesystemException) {
                continue;
            }

            if (! $present) {
                $this->transactions->run(fn (): bool => $this->works->ensureAnalysisDownloadLocked(
                    $work->int('document_id'),
                    ProcessUuid::derived('prepare-download-recovery:'.$work->string('id')),
                    $work->int('head_generation'),
                ));
            }
        }
    }

    public function allocate(int $documentId): ?ProcessUuid
    {
        if ($documentId < 1) {
            throw new \InvalidArgumentException('Document identity required.');
        }
        $intent = new ProcessUuid((string) Str::uuid());

        return $this->transactions->run(fn (): ?ProcessUuid => $this->works->allocateRevalidationLocked(
            documentId: $documentId,
            intentId: $intent,
        ));
    }
}

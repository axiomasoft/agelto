<?php

declare(strict_types=1);

namespace App\Services\Procurement\Prepare\Tools;

use App\Actions\Procurement\Document\MarkDocumentUnprocessableAction;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Enums\Procurement\Document\UnprocessableReason;
use App\Models\Procurement\Document\Document;
use App\Models\Procurement\Document\DocumentVersion;
use App\Services\Procurement\Prepare\RepresentationWriter;
use Closure;
use Illuminate\Contracts\Filesystem\Filesystem;
use RuntimeException;

/** Shared helpers for prepared representation storage paths and unprocessable marking across strategies. */
final class PreparedRepresentationHelper
{
    public static function preparedPath(DocumentVersion $version, string $suffix): string
    {
        return 'documents/'.substr($version->content_hash, 0, 2)."/{$version->content_hash}.prepared.{$suffix}";
    }

    public static function preparedPathForKind(DocumentVersion $version, RepresentationKind $kind): string
    {
        return self::preparedPath($version, "{$kind->value}.{$kind->extension()}");
    }

    public static function acceptsPdfFile(string $path): bool
    {
        if (is_link($path) || ! is_file($path)) {
            return false;
        }

        $size = @filesize($path);

        if (! is_int($size) || $size <= 0) {
            return false;
        }

        return @file_get_contents($path, false, null, 0, 4) === '%PDF';
    }

    /** @param Closure(): array<string, mixed> $meta */
    public static function writePdf(
        RepresentationWriter $writer,
        Filesystem $disk,
        DocumentVersion $version,
        string $diskName,
        string $localOutput,
        Closure $meta,
    ): void {
        $preparedPath = self::preparedPath($version, 'pdf');
        $pdfStream = fopen($localOutput, 'rb');

        if (! is_resource($pdfStream)) {
            throw new RuntimeException("Не удалось открыть PDF после конвертации: {$localOutput}");
        }

        try {
            $writer->writeStream(
                disk: $disk,
                version: $version,
                kind: RepresentationKind::Pdf,
                path: $preparedPath,
                stream: $pdfStream,
                attributes: [
                    'storage_path' => $preparedPath,
                    'disk' => $diskName,
                    'size_bytes' => (int) filesize($localOutput),
                    'mime' => 'application/pdf',
                    'meta' => $meta(),
                    'generated_at' => now(),
                ],
            );
        } finally {
            fclose($pdfStream);
        }
    }

    public static function markUnprocessable(
        MarkDocumentUnprocessableAction $action,
        Document $document,
        UnprocessableReason $reason,
        string $detail,
    ): void {
        $action->execute($document, $reason, $detail);
    }
}
